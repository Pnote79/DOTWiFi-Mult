<?php
/**
 * ==========================================================================
 * login_tracker.php — Pelacakan Perangkat (HP/PC), IP, Lokasi & Riwayat Login
 * Path              : db/login_tracker.php
 * ==========================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';

if (!function_exists('loginTrackerEnsureTable')) {
    function loginTrackerEnsureTable(?PDO $pdo = null): void
    {
        $pdo = $pdo ?? db();
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS user_login_logs (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id       INTEGER NOT NULL,
                username      TEXT NOT NULL DEFAULT '',
                role          TEXT NOT NULL DEFAULT '',
                ip_address    TEXT NOT NULL DEFAULT '',
                device_type   TEXT NOT NULL DEFAULT '',
                device_name   TEXT NOT NULL DEFAULT '',
                os_name       TEXT NOT NULL DEFAULT '',
                browser       TEXT NOT NULL DEFAULT '',
                user_agent    TEXT NOT NULL DEFAULT '',
                location      TEXT NOT NULL DEFAULT '',
                isp           TEXT NOT NULL DEFAULT '',
                latitude      REAL DEFAULT NULL,
                longitude     REAL DEFAULT NULL,
                router_status TEXT NOT NULL DEFAULT '',
                logged_in_at  DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ull_user_id ON user_login_logs (user_id, id DESC)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ull_ip ON user_login_logs (ip_address, id DESC)');
    }
}

if (!function_exists('loginTrackerClientIp')) {
    function loginTrackerClientIp(): string
    {
        $candidates = [
            $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
            $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '',
            $_SERVER['HTTP_X_REAL_IP'] ?? '',
            $_SERVER['REMOTE_ADDR'] ?? '',
        ];
        foreach ($candidates as $raw) {
            if (!is_string($raw) || trim($raw) === '') {
                continue;
            }
            foreach (explode(',', $raw) as $part) {
                $ip = trim($part);
                if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }
        return '0.0.0.0';
    }
}

if (!function_exists('loginTrackerIsPrivateIp')) {
    function loginTrackerIsPrivateIp(string $ip): bool
    {
        if ($ip === '' || $ip === '0.0.0.0' || $ip === '::1') {
            return true;
        }
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) === false;
    }
}

if (!function_exists('loginTrackerParseUa')) {
    /**
     * @return array{device_type: string, device_name: string, os_name: string, browser: string}
     */
    function loginTrackerParseUa(string $ua): array
    {
        $uaTrim = trim($ua);
        if ($uaTrim === '') {
            return [
                'device_type' => 'Tidak Diketahui',
                'device_name' => 'Perangkat Tidak Diketahui',
                'os_name'     => '-',
                'browser'     => '-',
            ];
        }

        // 1. OS Detection
        $osName = 'Lainnya';
        if (preg_match('/Android\s*([0-9.]+)?/i', $uaTrim, $m)) {
            $osName = 'Android' . (!empty($m[1]) ? ' ' . $m[1] : '');
        } elseif (preg_match('/iPhone OS ([0-9_]+)/i', $uaTrim, $m)) {
            $osName = 'iOS ' . str_replace('_', '.', $m[1]);
        } elseif (preg_match('/iPad;.*CPU OS ([0-9_]+)/i', $uaTrim, $m)) {
            $osName = 'iPadOS ' . str_replace('_', '.', $m[1]);
        } elseif (preg_match('/Windows NT 10\.0/i', $uaTrim)) {
            $osName = 'Windows 10/11';
        } elseif (preg_match('/Windows NT ([0-9.]+)/i', $uaTrim, $m)) {
            $osName = 'Windows (' . $m[1] . ')';
        } elseif (preg_match('/Mac OS X ([0-9_]+)/i', $uaTrim, $m)) {
            $osName = 'macOS ' . str_replace('_', '.', $m[1]);
        } elseif (stripos($uaTrim, 'Linux') !== false) {
            $osName = 'Linux';
        }

        // 2. Device Type & Model/Brand Detection
        $deviceType = 'PC / Laptop';
        $deviceName = $osName;

        if (preg_match('/iPhone/i', $uaTrim)) {
            $deviceType = 'HP (Mobile)';
            $deviceName = 'Apple iPhone';
        } elseif (preg_match('/iPad/i', $uaTrim)) {
            $deviceType = 'Tablet';
            $deviceName = 'Apple iPad';
        } elseif (stripos($uaTrim, 'Android') !== false) {
            $deviceType = (stripos($uaTrim, 'Mobile') !== false) ? 'HP (Mobile)' : 'Tablet / HP';
            $deviceName = 'HP Android';

            // Coba ekstrak model HP dari token (...) Android
            if (preg_match('/Android[^;)]*;\s*([^;)]+?)(?:\s+Build\/|\))/i', $uaTrim, $dm)) {
                $model = trim($dm[1]);
                $model = preg_replace('/^(?:wv|K|U|Linux)\s*;?\s*/i', '', $model) ?? $model;
                if ($model !== '' && strtoupper($model) !== 'K' && stripos($model, 'Linux') === false) {
                    $brandPrefix = '';
                    $upper = strtoupper($model);
                    if (str_starts_with($upper, 'SM-')) {
                        $brandPrefix = 'Samsung ';
                    } elseif (str_starts_with($upper, 'CPH') || str_starts_with($upper, 'P')) {
                        if (str_starts_with($upper, 'CPH')) $brandPrefix = 'OPPO ';
                    } elseif (str_starts_with($upper, 'RMX')) {
                        $brandPrefix = 'Realme ';
                    } elseif (str_starts_with($upper, 'V2') || str_starts_with($upper, 'V1') || stripos($model, 'vivo') !== false) {
                        if (stripos($model, 'vivo') === false && preg_match('/^V\d{4}/i', $model)) $brandPrefix = 'Vivo ';
                    } elseif (preg_match('/^(2\d{6}|M2\d|Redmi|POCO|Mi\s)/i', $model) && stripos($model, 'Xiaomi') === false) {
                        $brandPrefix = 'Xiaomi ';
                    } elseif (str_starts_with($upper, 'ASUS_')) {
                        $brandPrefix = 'ASUS ';
                    } elseif (str_starts_with($upper, 'INFINIX') || str_starts_with($upper, 'X6')) {
                        if (stripos($model, 'Infinix') === false && preg_match('/^X\d{3,4}/i', $model)) $brandPrefix = 'Infinix ';
                    }
                    $deviceName = $brandPrefix . $model;
                }
            }
        } elseif (preg_match('/Mobile|Opera Mini|IEMobile/i', $uaTrim)) {
            $deviceType = 'HP (Mobile)';
            $deviceName = 'Perangkat Mobile';
        } elseif (stripos($uaTrim, 'Windows') !== false) {
            $deviceName = 'PC / Laptop Windows';
        } elseif (stripos($uaTrim, 'Macintosh') !== false) {
            $deviceName = 'MacBook / iMac';
        } elseif (stripos($uaTrim, 'Linux') !== false) {
            $deviceName = 'PC / Laptop Linux';
        }

        // 3. Browser / App Detection
        $browser = 'Browser Lainnya';
        if (stripos($uaTrim, 'DOiTWiFi') !== false || stripos($uaTrim, 'KWHotspot') !== false) {
            $browser = 'Aplikasi Android DOiTWiFi';
        } elseif (preg_match('/EdgA?\/([0-9.]+)/i', $uaTrim, $bm)) {
            $browser = 'Microsoft Edge ' . explode('.', $bm[1])[0];
        } elseif (preg_match('/OPR\/([0-9.]+)/i', $uaTrim, $bm)) {
            $browser = 'Opera ' . explode('.', $bm[1])[0];
        } elseif (preg_match('/SamsungBrowser\/([0-9.]+)/i', $uaTrim, $bm)) {
            $browser = 'Samsung Internet ' . explode('.', $bm[1])[0];
        } elseif (preg_match('/MiuiBrowser\/([0-9.]+)/i', $uaTrim, $bm)) {
            $browser = 'Mi Browser ' . explode('.', $bm[1])[0];
        } elseif (preg_match('/Firefox\/([0-9.]+)/i', $uaTrim, $bm)) {
            $browser = 'Firefox ' . explode('.', $bm[1])[0];
        } elseif (preg_match('/CriOS\/([0-9.]+)/i', $uaTrim, $bm)) {
            $browser = 'Chrome iOS ' . explode('.', $bm[1])[0];
        } elseif (preg_match('/Chrome\/([0-9.]+)/i', $uaTrim, $bm)) {
            $isWv = (stripos($uaTrim, '; wv)') !== false || stripos($uaTrim, 'Version/') !== false);
            $browser = ($isWv ? 'Android WebView / Chrome ' : 'Chrome ') . explode('.', $bm[1])[0];
        } elseif (preg_match('/Version\/([0-9.]+).*Safari/i', $uaTrim, $bm)) {
            $browser = 'Safari ' . explode('.', $bm[1])[0];
        } elseif (stripos($uaTrim, 'Safari') !== false) {
            $browser = 'Safari';
        }

        return [
            'device_type' => $deviceType,
            'device_name' => mb_substr($deviceName, 0, 120),
            'os_name'     => mb_substr($osName, 0, 60),
            'browser'     => mb_substr($browser, 0, 80),
        ];
    }
}

if (!function_exists('loginTrackerGeoIp')) {
    /**
     * @return array{location: string, isp: string, latitude: ?float, longitude: ?float}
     */
    function loginTrackerGeoIp(string $ip, ?PDO $pdo = null): array
    {
        if (loginTrackerIsPrivateIp($ip)) {
            return [
                'location'  => 'Jaringan Lokal / LAN (' . $ip . ')',
                'isp'       => 'Lokal',
                'latitude'  => null,
                'longitude' => null,
            ];
        }

        $pdo = $pdo ?? db();
        // Cek cache 24 jam di tabel user_login_logs agar login cepat
        try {
            $st = $pdo->prepare("
                SELECT location, isp, latitude, longitude
                FROM user_login_logs
                WHERE ip_address = :ip
                  AND location != ''
                  AND location NOT LIKE 'IP Publik%'
                  AND logged_in_at >= datetime('now', '+7 hours', '-1 day')
                ORDER BY id DESC
                LIMIT 1
            ");
            $st->execute([':ip' => $ip]);
            $cached = $st->fetch(PDO::FETCH_ASSOC);
            if ($cached) {
                return [
                    'location'  => (string) $cached['location'],
                    'isp'       => (string) ($cached['isp'] ?? ''),
                    'latitude'  => $cached['latitude'] !== null ? (float) $cached['latitude'] : null,
                    'longitude' => $cached['longitude'] !== null ? (float) $cached['longitude'] : null,
                ];
            }
        } catch (Throwable) {
            // abaikan cache miss
        }

        $url = 'http://ip-api.com/json/' . rawurlencode($ip) . '?fields=status,country,regionName,city,isp,lat,lon';
        $raw = '';
        if (function_exists('curl_init')) {
            $ch = @curl_init($url);
            if ($ch) {
                @curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 1,
                    CURLOPT_TIMEOUT        => 2,
                ]);
                $resp = @curl_exec($ch);
                if (is_string($resp)) {
                    $raw = $resp;
                }
                @curl_close($ch);
            }
        } else {
            $ctx = stream_context_create(['http' => ['timeout' => 1.5]]);
            $resp = @file_get_contents($url, false, $ctx);
            if (is_string($resp)) {
                $raw = $resp;
            }
        }

        if ($raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json) && ($json['status'] ?? '') === 'success') {
                $parts = array_filter([
                    trim((string) ($json['city'] ?? '')),
                    trim((string) ($json['regionName'] ?? '')),
                    trim((string) ($json['country'] ?? '')),
                ], fn($v) => $v !== '');
                return [
                    'location'  => $parts ? implode(', ', $parts) : ('IP Publik (' . $ip . ')'),
                    'isp'       => trim((string) ($json['isp'] ?? '')),
                    'latitude'  => isset($json['lat']) ? (float) $json['lat'] : null,
                    'longitude' => isset($json['lon']) ? (float) $json['lon'] : null,
                ];
            }
        }

        return [
            'location'  => 'IP Publik (' . $ip . ')',
            'isp'       => '-',
            'latitude'  => null,
            'longitude' => null,
        ];
    }
}

if (!function_exists('loginTrackerReverseGeo')) {
    function loginTrackerReverseGeo(float $lat, float $lon): string
    {
        $url = 'https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat='
            . rawurlencode((string) $lat)
            . '&lon=' . rawurlencode((string) $lon)
            . '&zoom=14&addressdetails=1';
        $raw = '';
        if (function_exists('curl_init')) {
            $ch = @curl_init($url);
            if ($ch) {
                @curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 1,
                    CURLOPT_TIMEOUT        => 2,
                    CURLOPT_USERAGENT      => 'DOiTWiFi-Panel/1.0',
                ]);
                $resp = @curl_exec($ch);
                if (is_string($resp)) {
                    $raw = $resp;
                }
                @curl_close($ch);
            }
        } else {
            $ctx = stream_context_create([
                'http' => [
                    'timeout' => 1.5,
                    'header'  => "User-Agent: DOiTWiFi-Panel/1.0\r\n",
                ],
            ]);
            $resp = @file_get_contents($url, false, $ctx);
            if (is_string($resp)) {
                $raw = $resp;
            }
        }

        if ($raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                $addr = is_array($json['address'] ?? null) ? $json['address'] : [];
                $parts = array_filter([
                    trim((string) ($addr['village'] ?? $addr['suburb'] ?? $addr['neighbourhood'] ?? '')),
                    trim((string) ($addr['city_district'] ?? $addr['district'] ?? '')),
                    trim((string) ($addr['city'] ?? $addr['town'] ?? $addr['county'] ?? $addr['regency'] ?? '')),
                    trim((string) ($addr['state'] ?? '')),
                ], fn($v) => $v !== '');
                $parts = array_values(array_unique($parts));
                if ($parts) {
                    return implode(', ', array_slice($parts, 0, 3));
                }
                if (!empty($json['display_name'])) {
                    return mb_substr((string) $json['display_name'], 0, 120);
                }
            }
        }
        return sprintf('GPS (%.5f, %.5f)', $lat, $lon);
    }
}

if (!function_exists('loginTrackerRecord')) {
    function loginTrackerRecord(int $userId, string $username, string $role, bool $routerOnline = false): void
    {
        if ($userId <= 0) {
            return;
        }
        $pdo = db();
        loginTrackerEnsureTable($pdo);

        $ip  = loginTrackerClientIp();
        $ua  = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $dev = loginTrackerParseUa($ua);
        $geo = loginTrackerGeoIp($ip, $pdo);

        // Jika browser/HP mengirim koordinat GPS saat login, prioritaskan lokasi GPS yang lebih akurat
        $rawLat = $_POST['geo_lat'] ?? null;
        $rawLng = $_POST['geo_lng'] ?? null;
        if (is_numeric($rawLat) && is_numeric($rawLng)) {
            $gLat = (float) $rawLat;
            $gLng = (float) $rawLng;
            if ($gLat >= -90.0 && $gLat <= 90.0 && $gLng >= -180.0 && $gLng <= 180.0 && ($gLat !== 0.0 || $gLng !== 0.0)) {
                $acc = is_numeric($_POST['geo_acc'] ?? null) ? (int) round((float) $_POST['geo_acc']) : 0;
                $gpsLoc = loginTrackerReverseGeo($gLat, $gLng);
                $geo['latitude']  = $gLat;
                $geo['longitude'] = $gLng;
                $geo['location']  = $gpsLoc . ($acc > 0 ? " (GPS ±{$acc}m)" : ' (GPS)');
            }
        }

        $st = $pdo->prepare("
            INSERT INTO user_login_logs (
                user_id, username, role, ip_address,
                device_type, device_name, os_name, browser, user_agent,
                location, isp, latitude, longitude, router_status, logged_in_at
            ) VALUES (
                :uid, :uname, :role, :ip,
                :dtype, :dname, :os, :brw, :ua,
                :loc, :isp, :lat, :lon, :rst, datetime('now', '+7 hours')
            )
        ");
        $st->execute([
            ':uid'   => $userId,
            ':uname' => $username,
            ':role'  => $role,
            ':ip'    => $ip,
            ':dtype' => $dev['device_type'],
            ':dname' => $dev['device_name'],
            ':os'    => $dev['os_name'],
            ':brw'   => $dev['browser'],
            ':ua'    => mb_substr($ua, 0, 500),
            ':loc'   => $geo['location'],
            ':isp'   => $geo['isp'],
            ':lat'   => $geo['latitude'],
            ':lon'   => $geo['longitude'],
            ':rst'   => $routerOnline ? 'online' : 'offline',
        ]);

        // Simpan maksimal 30 riwayat login terakhir per user agar DB tetap ringan
        $pdo->prepare("
            DELETE FROM user_login_logs
            WHERE user_id = :uid
              AND id NOT IN (
                  SELECT id FROM user_login_logs WHERE user_id = :uid2 ORDER BY id DESC LIMIT 30
              )
        ")->execute([':uid' => $userId, ':uid2' => $userId]);
    }
}

if (!function_exists('loginTrackerUserDetail')) {
    function loginTrackerUserDetail(int $userId, int $historyLimit = 10): ?array
    {
        $pdo = db();
        loginTrackerEnsureTable($pdo);

        $stU = $pdo->prepare("
            SELECT u.id, u.username, u.role, u.phone, u.telegram, u.chat_id, u.balance,
                   u.is_active, u.router_id, u.is_superadmin, u.created_at,
                   r.name AS router_name, r.hotspot_dns AS router_brand, r.host AS router_host
            FROM users u
            LEFT JOIN mikrotik_devices r ON r.id = u.router_id
            WHERE u.id = :id
            LIMIT 1
        ");
        $stU->execute([':id' => $userId]);
        $user = $stU->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            return null;
        }

        $stCnt = $pdo->prepare('SELECT COUNT(*) FROM user_login_logs WHERE user_id = :id');
        $stCnt->execute([':id' => $userId]);
        $loginCount = (int) $stCnt->fetchColumn();

        $limit = max(1, min(30, $historyLimit));
        $stLog = $pdo->prepare("
            SELECT id, ip_address, device_type, device_name, os_name, browser, user_agent,
                   location, isp, latitude, longitude, router_status, logged_in_at
            FROM user_login_logs
            WHERE user_id = :id
            ORDER BY id DESC
            LIMIT {$limit}
        ");
        $stLog->execute([':id' => $userId]);
        $history = $stLog->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return [
            'user'        => $user,
            'login_count' => $loginCount,
            'latest'      => $history[0] ?? null,
            'history'     => $history,
        ];
    }
}

if (!function_exists('loginTrackerLatestMap')) {
    /**
     * Ambil info login terakhir untuk sekumpulan user_id sekaligus.
     *
     * @param int[] $userIds
     * @return array<int, array<string, mixed>>
     */
    function loginTrackerLatestMap(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($id) => $id > 0)));
        if (empty($ids)) {
            return [];
        }
        try {
            $pdo = db();
            loginTrackerEnsureTable($pdo);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $sql = "
                SELECT l.user_id, l.ip_address, l.device_name, l.location, l.latitude, l.longitude, l.logged_in_at
                FROM user_login_logs l
                INNER JOIN (
                    SELECT user_id, MAX(id) AS max_id
                    FROM user_login_logs
                    WHERE user_id IN ({$placeholders})
                    GROUP BY user_id
                ) m ON m.max_id = l.id
            ";
            $st = $pdo->prepare($sql);
            $st->execute($ids);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $out[(int) $row['user_id']] = $row;
            }
            return $out;
        } catch (Throwable) {
            return [];
        }
    }
}
