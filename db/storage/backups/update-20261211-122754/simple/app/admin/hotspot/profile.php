<?php
/**
 * ==========================================================================
 * profile.php — Manajemen Profil Paket Hotspot (MikroTik + SQLite Sync)
 * Path    : simple/app/admin/hotspot/profile.php
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../includes/routeros_api.class.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

function hsEsc(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Bangun script on-login MikroTik dinamis sesuai nama profile, harga jual,
 * harga modal/net admin, masa aktif, expired mode, dan lock MAC.
 */
function buildHotspotOnLogin(
    string $mtProfile,
    int $sellPrice,
    int $netPrice,
    string $validity,
    string $expMode = 'remc',
    string $lockMac = 'Enable'
): string {
    $expMode = in_array($expMode, ['remc', 'rem', 'ntfc', 'ntf'], true) ? $expMode : 'remc';
    $lockMac = ($lockMac === 'Disable') ? 'Disable' : 'Enable';
    $safeVal = str_replace(['"', ';', "\r", "\n"], '', trim($validity)) ?: '1d';
    $safePro = str_replace(['"', ';', "\r", "\n"], '', trim($mtProfile));

    $lockCmd = ($lockMac === 'Enable')
        ? ':local mac $"mac-address"; /ip hotspot user set mac-address=$mac [find where name=$user];'
        : '';

    $recordCmd = in_array($expMode, ['remc', 'ntfc'], true)
        ? ':local time [/system clock get time];'
            . ':local date [/system clock get date];'
            . ':local year [:pick $date 0 4];'
            . ':local month [:pick $date 5 7];'
            . ':local mac $"mac-address";'
            . ':local scriptname "$date-|-$time-|-$user-|-' . $netPrice . '-|-$address-|-$mac-|-' . $safeVal . '-|-' . $safePro . '-|-$comment";'
            . ':local owner "$month$year";'
            . '/system script add name=$scriptname owner=$owner source=$date comment="mikhmon";'
        : '';

    return ':put ",' . $expMode . ',' . $sellPrice . ',' . $safeVal . ',' . $netPrice . ',,' . $lockMac . ',";'
        . ':local comment [/ip hotspot user get [find where name=$user] comment];'
        . ':local ucode [:pick $comment 0 2];'
        . ':if ($ucode = "vc" or $ucode = "up" or $comment = "") do={'
        . ':local date [/system clock get date];'
        . ':local year [:pick $date 0 4];'
        . ':local month [:pick $date 5 7];'
        . '/system scheduler remove [find where name=$user];'
        . '/system scheduler add name=$user disable=no start-date=$date interval="' . $safeVal . '";'
        . ':delay 2s;'
        . ':local sid [/system scheduler find where name=$user];'
        . ':if ($sid != "") do={'
        . ':local exp [/system scheduler get $sid next-run];'
        . ':local getxp [:len $exp];'
        . ':if ($getxp = 15) do={'
        . ':local d [:pick $exp 0 6];'
        . ':local t [:pick $exp 7 16];'
        . ':local s "/";'
        . ':set exp "$d$s$year $t";'
        . '/ip hotspot user set comment=$exp [find where name=$user];'
        . '};'
        . ':if ($getxp = 8) do={'
        . '/ip hotspot user set comment="$date $exp" [find where name=$user];'
        . '};'
        . ':if ($getxp > 15) do={'
        . '/ip hotspot user set comment=$exp [find where name=$user];'
        . '};'
        . '};'
        . ':delay 1s;'
        . '/system scheduler remove [find where name=$user];'
        . $lockCmd
        . $recordCmd
        . '};';
}

/**
 * Bangun script on-event /system/scheduler monitoring user expired
 * secara dinamis sesuai nama profile MikroTik.
 */
function buildHotspotMonitorScript(string $mtProfile): string
{
    $safePro = str_replace(['"', ';', "\r", "\n"], '', trim($mtProfile));

    return ':local dateint do={:local montharray ( "jan","feb","mar","apr","may","jun","jul","aug","sep","oct","nov","dec" );'
        . ':local days [ :pick $d 4 6 ];'
        . ':local month [ :pick $d 0 3 ];'
        . ':local year [ :pick $d 7 11 ];'
        . ':local monthint ([ :find $montharray $month]);'
        . ':local month ($monthint + 1);'
        . ':if ( [len $month] = 1) do={:local zero ("0");:return [:tonum ("$year$zero$month$days")];} else={:return [:tonum ("$year$month$days")];}}; '
        . ':local timeint do={ :local hours [ :pick $t 0 2 ]; :local minutes [ :pick $t 3 5 ]; :return ($hours * 60 + $minutes) ; }; '
        . ':local date [ /system clock get date ]; '
        . ':local time [ /system clock get time ]; '
        . ':local today [$dateint d=$date] ; '
        . ':local curtime [$timeint t=$time] ; '
        . ':foreach i in [ /ip hotspot user find where profile="' . $safePro . '" ] do={ '
        . ':local comment [ /ip hotspot user get $i comment]; '
        . ':local name [ /ip hotspot user get $i name]; '
        . ':local gettime [:pic $comment 12 20]; '
        . ':if ([:pic $comment 3] = "/" and [:pic $comment 6] = "/") do={'
        . ':local expd [$dateint d=$comment] ; '
        . ':local expt [$timeint t=$gettime] ; '
        . ':if (($expd < $today and $expt < $curtime) or ($expd < $today and $expt > $curtime) or ($expd = $today and $expt < $curtime)) do={ '
        . '[ /ip hotspot user remove $i ]; [ /ip hotspot active remove [find where user=$name] ];}}}';
}

function parseHotspotOnLoginMeta(string $onLogin): array
{
    $meta = [
        'has_onlogin' => trim($onLogin) !== '',
        'exp_mode'    => 'remc',
        'lock_mac'    => 'Enable',
    ];
    if (preg_match('/:put\s+",([^,"]*),([^,"]*),([^,"]*),([^,"]*),([^,"]*),([^,"]*),"/', $onLogin, $m)) {
        $em = strtolower(trim($m[1]));
        if (in_array($em, ['remc', 'rem', 'ntfc', 'ntf', '0'], true)) {
            $meta['exp_mode'] = $em;
        }
        $lm = ucfirst(strtolower(trim($m[6])));
        if (in_array($lm, ['Enable', 'Disable'], true)) {
            $meta['lock_mac'] = $lm;
        }
    }
    return $meta;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken      = (string) $_SESSION['csrf_token'];
$successMessage = null;
$errorMessage   = null;
$warningMessage = null;

$connectRouter = static function (): RouterosAPI {
    $host = (defined('ROUTER_HOST') && trim((string) ROUTER_HOST) !== '') ? trim((string) ROUTER_HOST) : trim((string) ($_SESSION['router_ip'] ?? ''));
    $user = (defined('ROUTER_USER') && (string) ROUTER_USER !== '') ? (string) ROUTER_USER : (string) ($_SESSION['router_user'] ?? '');
    $pass = (defined('ROUTER_PASS') && (string) ROUTER_PASS !== '') ? (string) ROUTER_PASS : (string) ($_SESSION['router_pass'] ?? '');
    $port = (defined('ROUTER_PORT') && (int) ROUTER_PORT > 0) ? (int) ROUTER_PORT : (int) ($_SESSION['router_port'] ?? 8728);

    if ($host === '' || $user === '' || $pass === '') {
        throw new RuntimeException('Konfigurasi router MikroTik belum lengkap.');
    }

    $api           = new RouterosAPI();
    $api->debug    = false;
    $api->port     = $port > 0 ? $port : 8728;
    $api->timeout  = 5;
    $api->attempts = 1;

    if (!$api->connect($host, $user, $pass)) {
        $detail = $api->error_str ? (' — ' . $api->error_str) : '';
        throw new RuntimeException('Tidak dapat terhubung ke router MikroTik (' . $host . ':' . $api->port . ')' . $detail);
    }

    return $api;
};

$pdo = db();

/* ---------- AKSI POST: SIMPAN / HAPUS PROFIL ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    $action      = trim((string) ($_POST['action'] ?? ''));

    if (!hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif ($action === 'save_profile') {
        $dbId        = (int) ($_POST['db_id'] ?? 0);
        $mtId        = trim((string) ($_POST['mt_id'] ?? ''));
        $dispName    = trim((string) ($_POST['p_name'] ?? ''));
        $mtProfile   = preg_replace('/\s+/', '', trim((string) ($_POST['p_profile'] ?? ''))) ?? '';
        $rateLimit   = trim((string) ($_POST['p_simple'] ?? ''));
        $addrPool    = trim((string) ($_POST['ppool'] ?? 'none'));
        $sharedUsers = max(1, min(100, (int) ($_POST['shared_users'] ?? 1)));
        $validity    = trim((string) ($_POST['p_validity'] ?? '1d')) ?: '1d';
        $amount      = max(0, (int) ($_POST['p_price'] ?? 0));
        $margin      = max(0, (int) ($_POST['p_margin'] ?? 0));
        $length      = max(4, min(16, (int) ($_POST['p_length'] ?? 6)));
        $limitBytes  = max(0, (int) ($_POST['p_limitb'] ?? 0));
        $prefix      = preg_replace('/[^A-Za-z0-9\-_]/', '', trim((string) ($_POST['comment_prefix'] ?? ''))) ?? '';
        $expMode     = strtolower(trim((string) ($_POST['exp_mode'] ?? 'remc')));
        if (!in_array($expMode, ['remc', 'rem', 'ntfc', 'ntf', '0'], true)) {
            $expMode = 'remc';
        }
        $lockMac     = (trim((string) ($_POST['lock_mac'] ?? 'Enable')) === 'Disable') ? 'Disable' : 'Enable';
        $writeScript = !empty($_POST['write_onlogin']);

        if ($dispName === '' || $mtProfile === '') {
            $errorMessage = 'Nama tampilan voucher dan nama profile MikroTik wajib diisi.';
        } else {
            // 1. Simpan ke SQLite tabel profiles
            $dbOk = false;
            try {
                if ($dbId <= 0) {
                    $stFind = $pdo->prepare("SELECT id FROM profiles WHERE type = 'hotspot' AND profile = :p LIMIT 1");
                    $stFind->execute([':p' => $mtProfile]);
                    $dbId = (int) ($stFind->fetchColumn() ?: 0);
                }

                if ($dbId > 0) {
                    $stUp = $pdo->prepare(
                        "UPDATE profiles
                         SET name = :name, profile = :profile, validity = :validity,
                             amount = :amount, margin = :margin, length = :length,
                             limit_bytes = :limit_bytes, comment_prefix = :prefix, p_simple = :simple
                         WHERE id = :id"
                    );
                    $stUp->execute([
                        ':name'        => $dispName,
                        ':profile'     => $mtProfile,
                        ':validity'    => $validity,
                        ':amount'      => $amount,
                        ':margin'      => $margin,
                        ':length'      => $length,
                        ':limit_bytes' => $limitBytes,
                        ':prefix'      => $prefix,
                        ':simple'      => $rateLimit,
                        ':id'          => $dbId,
                    ]);
                } else {
                    $stIn = $pdo->prepare(
                        "INSERT INTO profiles
                            (type, name, profile, validity, amount, margin, quantity, length, limit_bytes, comment_prefix, p_simple)
                         VALUES
                            ('hotspot', :name, :profile, :validity, :amount, :margin, 1, :length, :limit_bytes, :prefix, :simple)"
                    );
                    $stIn->execute([
                        ':name'        => $dispName,
                        ':profile'     => $mtProfile,
                        ':validity'    => $validity,
                        ':amount'      => $amount,
                        ':margin'      => $margin,
                        ':length'      => $length,
                        ':limit_bytes' => $limitBytes,
                        ':prefix'      => $prefix,
                        ':simple'      => $rateLimit,
                    ]);
                }
                $dbOk = true;
            } catch (Throwable $e) {
                error_log('Profile DB save error: ' . $e->getMessage());
                $errorMessage = 'Gagal menyimpan ke database: ' . $e->getMessage();
            }

            // 2. Sinkron ke MikroTik
            if ($dbOk) {
                $mtSynced = false;
                $mtErr    = '';
                $api      = null;
                try {
                    $api = $connectRouter();
                    $mtParams = [
                        'name'               => $mtProfile,
                        'shared-users'       => (string) $sharedUsers,
                        'address-pool'       => $addrPool !== '' ? $addrPool : 'none',
                        'status-autorefresh' => '1m',
                    ];
                    if ($rateLimit !== '') {
                        $mtParams['rate-limit'] = $rateLimit;
                    }
                    if ($writeScript && strtolower($mtProfile) !== 'default') {
                        if ($expMode === '0') {
                            $mtParams['on-login'] = '';
                        } else {
                            $netPrice             = ($margin > 0) ? $margin : $amount;
                            $mtParams['on-login'] = buildHotspotOnLogin(
                                $mtProfile,
                                $amount,
                                $netPrice,
                                $validity,
                                $expMode,
                                $lockMac
                            );
                        }
                    }

                    // Cek apakah profile sudah ada di MikroTik
                    $foundId = $mtId;
                    if ($foundId === '') {
                        $existing = $api->comm('/ip/hotspot/user/profile/print', ['?name' => $mtProfile]);
                        if (is_array($existing) && !empty($existing[0]['.id'])) {
                            $foundId = (string) $existing[0]['.id'];
                        }
                    }

                    if ($foundId !== '') {
                        $mtParams['.id'] = $foundId;
                        $api->comm('/ip/hotspot/user/profile/set', $mtParams);
                    } else {
                        $api->comm('/ip/hotspot/user/profile/add', $mtParams);
                    }

                    // Sinkron System Scheduler monitoring (comment=MON-$profile)
                    $schName = 'MON-' . $mtProfile;
                    if ($writeScript && strtolower($mtProfile) !== 'default') {
                        $existingSch = $api->comm('/system/scheduler/print', ['?name' => $schName]);
                        if (!is_array($existingSch) || empty($existingSch[0]['.id'])) {
                            $existingSch = $api->comm('/system/scheduler/print', ['?comment' => $schName]);
                        }
                        $schId = (is_array($existingSch) && !empty($existingSch[0]['.id']))
                            ? (string) $existingSch[0]['.id']
                            : '';

                        if ($expMode === '0') {
                            if ($schId !== '') {
                                $api->comm('/system/scheduler/remove', ['.id' => $schId]);
                            }
                        } else {
                            $schParams = [
                                'name'       => $schName,
                                'comment'    => $schName,
                                'start-time' => '00:01:00',
                                'interval'   => '00:05:00',
                                'on-event'   => buildHotspotMonitorScript($mtProfile),
                            ];
                            if ($schId !== '') {
                                $schParams['.id'] = $schId;
                                $api->comm('/system/scheduler/set', $schParams);
                            } else {
                                $api->comm('/system/scheduler/add', $schParams);
                            }
                        }
                    }

                    $mtSynced = true;
                } catch (Throwable $e) {
                    $mtErr = $e->getMessage();
                    error_log('Profile MT sync error: ' . $mtErr);
                } finally {
                    if ($api instanceof RouterosAPI) {
                        $api->disconnect();
                    }
                }

                if ($mtSynced) {
                    $successMessage = "Profil \"{$dispName}\" ({$mtProfile}) berhasil disimpan ke Database & MikroTik"
                        . ($writeScript && $expMode !== '0' && strtolower($mtProfile) !== 'default'
                            ? " (+ on-login & scheduler MON-{$mtProfile})."
                            : '.');
                } else {
                    $warningMessage = "Profil \"{$dispName}\" tersimpan di Database, namun sinkron MikroTik gagal: {$mtErr}";
                }
            }
        }
    } elseif ($action === 'delete_profile') {
        $dbId   = (int) ($_POST['db_id'] ?? 0);
        $mtId   = trim((string) ($_POST['mt_id'] ?? ''));
        $mtName = trim((string) ($_POST['mt_name'] ?? ''));

        if (strtolower($mtName) === 'default') {
            $errorMessage = 'Profile bawaan "default" MikroTik tidak boleh dihapus.';
        } else {
            try {
                if ($dbId > 0) {
                    $stDel = $pdo->prepare("DELETE FROM profiles WHERE id = :id AND type = 'hotspot'");
                    $stDel->execute([':id' => $dbId]);
                } elseif ($mtName !== '') {
                    $stDel = $pdo->prepare("DELETE FROM profiles WHERE profile = :p AND type = 'hotspot'");
                    $stDel->execute([':p' => $mtName]);
                }

                $mtDeleted = false;
                if ($mtId !== '') {
                    $api = null;
                    try {
                        $api = $connectRouter();
                        $api->comm('/ip/hotspot/user/profile/remove', ['.id' => $mtId]);
                        if ($mtName !== '') {
                            $schName     = 'MON-' . $mtName;
                            $existingSch = $api->comm('/system/scheduler/print', ['?name' => $schName]);
                            if (!is_array($existingSch) || empty($existingSch[0]['.id'])) {
                                $existingSch = $api->comm('/system/scheduler/print', ['?comment' => $schName]);
                            }
                            if (is_array($existingSch) && !empty($existingSch[0]['.id'])) {
                                $api->comm('/system/scheduler/remove', ['.id' => (string) $existingSch[0]['.id']]);
                            }
                        }
                        $mtDeleted = true;
                    } catch (Throwable $e) {
                        $warningMessage = "Data dihapus dari Database, tetapi gagal menghapus dari MikroTik: " . $e->getMessage();
                    } finally {
                        if ($api instanceof RouterosAPI) {
                            $api->disconnect();
                        }
                    }
                }

                if ($warningMessage === null) {
                    $successMessage = sprintf(
                        'Profil %s berhasil dihapus%s.',
                        $mtName ?: ('#' . $dbId),
                        $mtDeleted ? ' dari Database & MikroTik' : ' dari Database'
                    );
                }
            } catch (Throwable $e) {
                $errorMessage = 'Gagal menghapus profil: ' . $e->getMessage();
            }
        }
    }
}

/* ---------- AMBIL DATA PROFIL (DB + MIKROTIK) ---------- */
$dbProfiles = [];
try {
    $rowsDb = $pdo->query(
        "SELECT id, name, profile, validity, amount, margin, length, limit_bytes, comment_prefix, p_simple
         FROM profiles
         WHERE type = 'hotspot'
         ORDER BY amount ASC, name ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rowsDb as $r) {
        $key = trim((string) ($r['profile'] ?? ''));
        if ($key !== '') {
            $dbProfiles[$key] = $r;
        }
    }
} catch (Throwable $e) {
    error_log('Load DB profiles error: ' . $e->getMessage());
}

$mtProfiles   = [];
$mtSchedulers = [];
$pools        = [];
$mtOnline     = false;
$api          = null;

try {
    $api = $connectRouter();
    $mtOnline = true;

    $rawMt = $api->comm('/ip/hotspot/user/profile/print', [
        '.proplist' => '.id,name,rate-limit,address-pool,shared-users,session-timeout,on-login',
    ]);
    if (is_array($rawMt)) {
        foreach ($rawMt as $p) {
            $nm = trim((string) ($p['name'] ?? ''));
            if ($nm !== '') {
                $mtProfiles[$nm] = $p;
            }
        }
    }

    $rawPool = $api->comm('/ip/pool/print', ['.proplist' => 'name']);
    if (is_array($rawPool)) {
        foreach ($rawPool as $pl) {
            $pn = trim((string) ($pl['name'] ?? ''));
            if ($pn !== '') {
                $pools[] = $pn;
            }
        }
    }

    $rawSch = $api->comm('/system/scheduler/print', ['.proplist' => '.id,name,comment,interval']);
    if (is_array($rawSch)) {
        foreach ($rawSch as $sc) {
            $sn = trim((string) ($sc['name'] ?? ''));
            $cm = trim((string) ($sc['comment'] ?? ''));
            if ($sn !== '') {
                $mtSchedulers[$sn] = $sc;
            }
            if ($cm !== '') {
                $mtSchedulers[$cm] = $sc;
            }
        }
    }
} catch (Throwable $e) {
    error_log('Load MT profiles error: ' . $e->getMessage());
    if ($errorMessage === null) {
        $warningMessage = $warningMessage ?? ('Router MikroTik tidak terjangkau — menampilkan profil dari database lokal. (' . $e->getMessage() . ')');
    }
} finally {
    if ($api instanceof RouterosAPI) {
        $api->disconnect();
    }
}

// Gabungkan seluruh profil dari MikroTik + Database
$allKeys = array_unique(array_merge(array_keys($dbProfiles), array_keys($mtProfiles)));
$merged  = [];

foreach ($allKeys as $profName) {
    $db = $dbProfiles[$profName] ?? null;
    $mt = $mtProfiles[$profName] ?? null;

    $amount = (int) ($db['amount'] ?? 0);
    $margin = (int) ($db['margin'] ?? 0);
    $profit = ($amount > 0 && $margin > 0) ? max(0, $amount - $margin) : 0;

    $syncState = ($db && $mt) ? 'synced' : ($mt ? 'mt_only' : 'db_only');
    $onLogMeta = parseHotspotOnLoginMeta((string) ($mt['on-login'] ?? ''));
    $hasSch    = isset($mtSchedulers['MON-' . $profName]);

    $merged[] = [
        'db_id'          => (int) ($db['id'] ?? 0),
        'mt_id'          => (string) ($mt['.id'] ?? ''),
        'profile'        => $profName,
        'display_name'   => trim((string) ($db['name'] ?? '')) ?: $profName,
        'validity'       => trim((string) ($db['validity'] ?? '')) ?: (trim((string) ($mt['session-timeout'] ?? '')) ?: 'Unlimited'),
        'amount'         => $amount,
        'margin'         => $margin,
        'profit'         => $profit,
        'limit_bytes'    => (int) ($db['limit_bytes'] ?? 0),
        'length'         => (int) ($db['length'] ?? 6) ?: 6,
        'comment_prefix' => trim((string) ($db['comment_prefix'] ?? '')),
        'rate_limit'     => trim((string) ($mt['rate-limit'] ?? '')) ?: trim((string) ($db['p_simple'] ?? '')),
        'address_pool'   => trim((string) ($mt['address-pool'] ?? 'none')) ?: 'none',
        'shared_users'   => (int) ($mt['shared-users'] ?? 1) ?: 1,
        'has_onlogin'    => $onLogMeta['has_onlogin'],
        'has_scheduler'  => $hasSch,
        'exp_mode'       => $onLogMeta['exp_mode'],
        'lock_mac'       => $onLogMeta['lock_mac'],
        'sync'           => $syncState,
    ];
}

// Urutkan berdasarkan harga jual (yang punya harga di atas, lalu nama)
usort($merged, static function (array $a, array $b): int {
    $ha = $a['amount'] > 0 ? 0 : 1;
    $hb = $b['amount'] > 0 ? 0 : 1;
    if ($ha !== $hb) {
        return $ha <=> $hb;
    }
    if ($a['amount'] !== $b['amount']) {
        return $a['amount'] <=> $b['amount'];
    }
    return strcasecmp($a['profile'], $b['profile']);
});

$totalAll    = count($merged);
$totalSynced = count(array_filter($merged, static fn($r) => $r['sync'] === 'synced'));
$totalReady  = count(array_filter($merged, static fn($r) => $r['db_id'] > 0 && $r['amount'] > 0));
$profits     = array_values(array_filter(array_column($merged, 'profit'), static fn($v) => $v > 0));
$avgProfit   = count($profits) > 0 ? (int) round(array_sum($profits) / count($profits)) : 0;

$routerName = (defined('ROUTER_NAME') && ROUTER_NAME !== '') ? ROUTER_NAME : (defined('ROUTER_HOST') ? ROUTER_HOST : 'MikroTik');

$pageTitle = 'Profil Paket Hotspot';
$bodyClass = 'light';

$pageCss = 'css/hotspot-profile.css';
include __DIR__ . '/../../../partials/layout.php';
?>

<header class="hs-topbar">
    <div class="hs-title-group">
        <h1>🎛️ Profil Paket Hotspot</h1>
        <span class="hs-chip"><?= $mtOnline ? '🟢 ' . hsEsc($routerName) : '🟠 Mode DB Lokal' ?></span>
    </div>
    <div class="hs-nav">
        <a href="<?= hsEsc(URL_HOTSPOT_ACTIVE) ?>" class="hs-pill">⚡ User Aktif</a>
        <a href="<?= hsEsc(URL_HOTSPOT_USER) ?>" class="hs-pill">🎟️ User</a>
        <a href="<?= hsEsc(URL_HOTSPOT_PROFILE) ?>" class="hs-pill active">🎛️ Profil</a>
        <a href="<?= hsEsc(URL_HOTSPOT_HOST) ?>" class="hs-pill">🖥️ Host</a>
        <a href="<?= hsEsc(URL_HOTSPOT_BINDING) ?>" class="hs-pill">🔗 Binding</a>
        <button type="button" class="hs-pill primary" onclick="openAddProfile()">＋ Tambah Profil</button>
        <button type="button" class="hs-pill" id="btn-theme" onclick="toggleHsTheme()">🌙 Gelap</button>
    </div>
</header>

<div class="hs-wrap">
    <?php if ($successMessage !== null): ?>
        <div class="hs-alert success" role="alert"><span>✅ <?= hsEsc($successMessage) ?></span></div>
    <?php endif; ?>
    <?php if ($warningMessage !== null): ?>
        <div class="hs-alert warn" role="alert"><span>⚠️ <?= hsEsc($warningMessage) ?></span></div>
    <?php endif; ?>
    <?php if ($errorMessage !== null): ?>
        <div class="hs-alert error" role="alert"><span>❌ <?= hsEsc($errorMessage) ?></span></div>
    <?php endif; ?>

    <!-- 4 KARTU KPI -->
    <section class="kpi-grid">
        <button type="button" class="kpi-card c-all" onclick="setSyncFilter('all')">
            <div class="kpi-lbl">Total Profil</div>
            <div class="kpi-val"><?= $totalAll ?></div>
            <div class="kpi-sub">Gabungan MikroTik &amp; DB</div>
        </button>
        <button type="button" class="kpi-card c-sync" onclick="setSyncFilter('synced')">
            <div class="kpi-lbl">Tersinkron DB+MT</div>
            <div class="kpi-val"><?= $totalSynced ?></div>
            <div class="kpi-sub">Aktif di router &amp; portal</div>
        </button>
        <button type="button" class="kpi-card c-ready" onclick="setSyncFilter('priced')">
            <div class="kpi-lbl">Siap Jual (Berharga)</div>
            <div class="kpi-val"><?= $totalReady ?></div>
            <div class="kpi-sub">Tampil di Seller &amp; QRIS</div>
        </button>
        <div class="kpi-card c-prof" style="cursor:default;">
            <div class="kpi-lbl">Rata-rata Profit</div>
            <div class="kpi-val">Rp <?= number_format($avgProfit, 0, ',', '.') ?></div>
            <div class="kpi-sub">Selisih harga jual &amp; modal</div>
        </div>
    </section>

    <!-- PANEL PROFIL -->
    <section class="hs-panel">
        <div class="hs-toolbar">
            <input type="search" id="q" class="hs-input" placeholder="🔍 Cari nama paket, profile MikroTik, kecepatan, atau masa aktif..." autocomplete="off">
            <div class="hs-nav">
                <button type="button" class="hs-pill active" data-sf="all">Semua (<?= $totalAll ?>)</button>
                <button type="button" class="hs-pill" data-sf="synced">Tersinkron (<?= $totalSynced ?>)</button>
                <button type="button" class="hs-pill" data-sf="unsynced">Belum Sinkron (<?= max(0, $totalAll - $totalSynced) ?>)</button>
            </div>
        </div>

        <div class="hs-table-wrap">
            <table class="hs-table">
                <thead>
                    <tr>
                        <th>Paket &amp; Profile MikroTik</th>
                        <th>Masa Aktif</th>
                        <th>Harga Jual / Modal</th>
                        <th>Kuota &amp; Shared</th>
                        <th>Kode Voucher</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($merged as $p):
                        $syncLabel = match ($p['sync']) {
                            'synced'  => '✓ DB + MT',
                            'mt_only' => 'MT Only',
                            default   => 'DB Only',
                        };
                    ?>
                        <tr class="prof-row"
                            data-sync="<?= hsEsc($p['sync']) ?>"
                            data-priced="<?= ($p['db_id'] > 0 && $p['amount'] > 0) ? 'yes' : 'no' ?>"
                            data-search="<?= hsEsc(strtolower($p['display_name'] . ' ' . $p['profile'] . ' ' . $p['rate_limit'] . ' ' . $p['validity'])) ?>">
                            <td>
                                <span class="p-title"><?= hsEsc($p['display_name']) ?></span>
                                <span class="p-sub">
                                    <span class="mono-chip"><?= hsEsc($p['profile']) ?></span>
                                    <?php if ($p['rate_limit'] !== ''): ?>
                                        <span>⚡ <?= hsEsc($p['rate_limit']) ?></span>
                                    <?php endif; ?>
                                    <span class="sync-pill <?= hsEsc($p['sync']) ?>"><?= $syncLabel ?></span>
                                    <?php if (!empty($p['has_onlogin'])): ?>
                                        <span class="sync-pill synced" title="Script on-login aktif (<?= hsEsc($p['exp_mode']) ?> · MAC <?= hsEsc($p['lock_mac']) ?>)">⚡ On-Login</span>
                                    <?php endif; ?>
                                    <?php if (!empty($p['has_scheduler'])): ?>
                                        <span class="sync-pill synced" title="System Scheduler monitoring aktif (MON-<?= hsEsc($p['profile']) ?>)">⏱ MON-<?= hsEsc($p['profile']) ?></span>
                                    <?php endif; ?>
                                </span>
                            </td>
                            <td>
                                <span class="val-pill">⏱ <?= hsEsc($p['validity']) ?></span>
                            </td>
                            <td>
                                <?php if ($p['amount'] > 0): ?>
                                    <span class="price-main">Rp <?= number_format($p['amount'], 0, ',', '.') ?></span>
                                    <span class="price-sub">
                                        Modal: Rp <?= number_format($p['margin'], 0, ',', '.') ?>
                                        <?php if ($p['profit'] > 0): ?>
                                            · <span class="profit-tag">+Rp <?= number_format($p['profit'], 0, ',', '.') ?></span>
                                        <?php endif; ?>
                                    </span>
                                <?php else: ?>
                                    <span style="color:var(--hs-muted);font-size:.8rem;">Belum diatur</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span style="font-weight:700;display:block;"><?= $p['limit_bytes'] > 0 ? $p['limit_bytes'] . ' GB' : 'Unlimited' ?></span>
                                <span class="price-sub">👥 <?= $p['shared_users'] ?> User · Pool: <?= hsEsc($p['address_pool']) ?></span>
                            </td>
                            <td>
                                <span class="mono-chip"><?= $p['length'] ?> digit</span>
                                <?php if ($p['comment_prefix'] !== ''): ?>
                                    <span class="price-sub">Prefix: <?= hsEsc($p['comment_prefix']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="act-row">
                                    <button type="button" class="btn-act btn-ed"
                                            onclick='openEditProfile(<?= htmlspecialchars((string) json_encode($p, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>)'>
                                        ✏️ Edit
                                    </button>
                                    <?php if (strtolower($p['profile']) !== 'default'): ?>
                                        <form method="post" class="del-form" data-name="<?= hsEsc($p['display_name'] . ' (' . $p['profile'] . ')') ?>">
                                            <input type="hidden" name="csrf_token" value="<?= hsEsc($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete_profile">
                                            <input type="hidden" name="db_id" value="<?= $p['db_id'] ?>">
                                            <input type="hidden" name="mt_id" value="<?= hsEsc($p['mt_id']) ?>">
                                            <input type="hidden" name="mt_name" value="<?= hsEsc($p['profile']) ?>">
                                            <button type="submit" class="btn-act btn-del" title="Hapus profil">🗑️</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <tr id="emptyRow" style="<?= count($merged) > 0 ? 'display:none;' : '' ?>">
                        <td colspan="6" class="empty-cell">Belum ada profil hotspot. Klik <b>＋ Tambah Profil</b> untuk membuat paket pertama.</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
</div>

<!-- MODAL TAMBAH / EDIT PROFIL -->
<div class="modal fade" id="modalProfile" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="post" class="modal-content">
            <div class="modal-header py-3">
                <h5 class="modal-title" id="modalTitle" style="font-weight:800;font-size:1rem;">🎛️ Form Profil Hotspot</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Tutup" style="color:var(--hs-muted);">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= hsEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="save_profile">
                <input type="hidden" name="db_id" id="f_db_id" value="0">
                <input type="hidden" name="mt_id" id="f_mt_id" value="">

                <div class="form-row">
                    <div class="col-12 form-group">
                        <label for="f_name">Nama Paket / Voucher (Tampilan Portal &amp; Seller)</label>
                        <input type="text" name="p_name" id="f_name" class="form-control" placeholder="Contoh: 1 Hari 5K" required>
                    </div>
                    <div class="col-6 form-group">
                        <label for="f_profile">Nama Profile MikroTik (Tanpa Spasi)</label>
                        <input type="text" name="p_profile" id="f_profile" class="form-control" placeholder="Contoh: 5K-1HARI" required>
                    </div>
                    <div class="col-6 form-group">
                        <label for="f_simple">Rate Limit (Upload/Download)</label>
                        <input type="text" name="p_simple" id="f_simple" class="form-control" placeholder="Contoh: 2M/5M">
                    </div>

                    <div class="col-4 form-group">
                        <label for="f_validity">Masa Aktif</label>
                        <input type="text" name="p_validity" id="f_validity" class="form-control" placeholder="1d / 6h / 30d" required>
                    </div>
                    <div class="col-4 form-group">
                        <label for="f_shared">Shared Users</label>
                        <input type="number" name="shared_users" id="f_shared" class="form-control" min="1" max="100" value="1">
                    </div>
                    <div class="col-4 form-group">
                        <label for="f_pool">Address Pool</label>
                        <select name="ppool" id="f_pool" class="form-control">
                            <option value="none">none</option>
                            <?php foreach ($pools as $pl): ?>
                                <option value="<?= hsEsc($pl) ?>"><?= hsEsc($pl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-6 form-group">
                        <label for="f_price">Harga Jual (Rp)</label>
                        <input type="number" name="p_price" id="f_price" class="form-control" min="0" step="500" value="0" required>
                    </div>
                    <div class="col-6 form-group">
                        <label for="f_margin">Harga Modal Seller (Rp)</label>
                        <input type="number" name="p_margin" id="f_margin" class="form-control" min="0" step="500" value="0">
                    </div>

                    <div class="col-12 form-group">
                        <div class="profit-preview">
                            <span>Estimasi Profit Seller / Voucher</span>
                            <span id="profitVal">Rp 0</span>
                        </div>
                    </div>

                    <div class="col-4 form-group">
                        <label for="f_limitb">Kuota (GB, 0=Unl)</label>
                        <input type="number" name="p_limitb" id="f_limitb" class="form-control" min="0" value="0">
                    </div>
                    <div class="col-4 form-group">
                        <label for="f_length">Panjang Kode</label>
                        <input type="number" name="p_length" id="f_length" class="form-control" min="4" max="16" value="6">
                    </div>
                    <div class="col-4 form-group">
                        <label for="f_prefix">Prefix (Opsional)</label>
                        <input type="text" name="comment_prefix" id="f_prefix" class="form-control" maxlength="3" placeholder="Kosongkan">
                    </div>

                    <div class="col-6 form-group mb-2">
                        <label for="f_expmode">Expired Mode (On-Login)</label>
                        <select name="exp_mode" id="f_expmode" class="form-control">
                            <option value="remc">remc — Remove &amp; Record Mikhmon</option>
                            <option value="rem">rem — Remove Only</option>
                            <option value="ntfc">ntfc — Notice &amp; Record Mikhmon</option>
                            <option value="ntf">ntf — Notice Only</option>
                            <option value="0">0 — Tanpa Script On-Login</option>
                        </select>
                    </div>
                    <div class="col-6 form-group mb-2">
                        <label for="f_lockmac">Lock MAC Address</label>
                        <select name="lock_mac" id="f_lockmac" class="form-control">
                            <option value="Enable">Enable (Kunci 1 Perangkat)</option>
                            <option value="Disable">Disable (Bebas Ganti HP)</option>
                        </select>
                    </div>
                    <div class="col-12 form-group mb-0">
                        <div class="custom-control custom-checkbox mb-1">
                            <input type="checkbox" class="custom-control-input" id="f_write_onlogin" name="write_onlogin" value="1" checked>
                            <label class="custom-control-label" for="f_write_onlogin" style="font-size:.78rem;">
                                Tulis script <code>on-login</code> &amp; system scheduler (<code>MON-$profile</code>) dinamis ke MikroTik
                            </label>
                        </div>
                        <div id="onLoginPreview" style="font-family:monospace;font-size:.71rem;color:var(--hs-muted);background:var(--hs-soft);border:1px dashed var(--hs-border);border-radius:8px;padding:7px 9px;word-break:break-all;"></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-primary font-weight-bold px-3">💾 Simpan &amp; Sinkron</button>
            </div>
        </form>
    </div>
</div>

</div><!-- /#main-content -->

<script src="<?= htmlspecialchars(backend_asset('js/hotspot-profile.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
