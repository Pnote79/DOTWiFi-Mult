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
require_once __DIR__ . '/../../../../db/income_logs.php';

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
 * Pecah string rate-limit MikroTik menjadi parameter /queue simple.
 * Format penuh: "rx/tx [brx/btx] [thrx/thtx] [trx/ttx] [prio] [lminrx/lmintx]"
 */
function parseSimpleQueueRateLimit(string $rateLimit): array
{
    $clean = trim(preg_replace('/\s+/', ' ', str_replace(['"', ';', "\r", "\n"], '', $rateLimit)) ?? '');
    if ($clean === '') {
        return [
            'max-limit'       => '3M/5M',
            'burst-limit'     => '10M/15M',
            'burst-threshold' => '3M/5M',
            'burst-time'      => '50s/50s',
            'priority'        => '8/8',
            'limit-at'        => '1M/1M',
        ];
    }

    $parts = explode(' ', $clean);
    $burstTime = $parts[3] ?? '';
    if ($burstTime !== '' && preg_match('/^\d+\/\d+$/', $burstTime)) {
        [$btUp, $btDn] = explode('/', $burstTime);
        $burstTime = $btUp . 's/' . $btDn . 's';
    }
    $prio = $parts[4] ?? '';
    if ($prio !== '' && ctype_digit($prio)) {
        $prio = $prio . '/' . $prio;
    }
    return [
        'max-limit'       => $parts[0] ?? '',
        'burst-limit'     => $parts[1] ?? '',
        'burst-threshold' => $parts[2] ?? '',
        'burst-time'      => $burstTime,
        'priority'        => $prio,
        'limit-at'        => $parts[5] ?? '',
    ];
}

/**
 * Bangun fragmen argumen /queue simple add dari rate-limit, parent, dan queue-type.
 */
function buildSimpleQueueArgs(string $rateLimit, string $queueParent, string $queueType): string
{
    $rl     = parseSimpleQueueRateLimit($rateLimit);
    $parent = str_replace(['"', ';', "\r", "\n"], '', trim($queueParent));
    $qType  = str_replace(['"', ';', "\r", "\n"], '', trim($queueType));

    $args = [];
    if ($qType !== '') {
        $args[] = 'queue="' . $qType . '"';
    }
    if ($rl['burst-limit'] !== '') {
        $args[] = 'burst-limit="' . $rl['burst-limit'] . '"';
    }
    if ($rl['burst-threshold'] !== '') {
        $args[] = 'burst-threshold="' . $rl['burst-threshold'] . '"';
    }
    if ($rl['burst-time'] !== '') {
        $args[] = 'burst-time="' . $rl['burst-time'] . '"';
    }
    if ($rl['max-limit'] !== '') {
        $args[] = 'max-limit="' . $rl['max-limit'] . '"';
    }
    if ($rl['limit-at'] !== '') {
        $args[] = 'limit-at="' . $rl['limit-at'] . '"';
    }
    if ($rl['priority'] !== '') {
        $args[] = 'priority="' . $rl['priority'] . '"';
    }
    if ($parent !== '' && strtolower($parent) !== 'none') {
        $args[] = 'parent="' . $parent . '"';
    }
    return implode(' ', $args);
}

/**
 * Bangun script on-login MikroTik dinamis sesuai nama profile, harga jual,
 * harga modal/net admin, masa aktif, expired mode, lock MAC, dan opsi binding.
 */
function buildHotspotOnLogin(
    string $mtProfile,
    int $sellPrice,
    int $netPrice,
    string $validity,
    string $expMode = 'remc',
    string $lockMac = 'Enable',
    bool $autoBinding = false,
    string $rateLimit = '',
    string $queueParent = '4.HOTSPOT',
    string $queueType = 'hotspot cake/hotspot cake',
    string $logTarget = 'both',
    string $ingestUrl = '',
    string $ingestToken = '',
    int $routerId = 0
): string {
    $expMode   = in_array($expMode, ['remc', 'rem', 'ntfc', 'ntf'], true) ? $expMode : 'remc';
    $lockMac   = ($lockMac === 'Disable') ? 'Disable' : 'Enable';
    $logTarget = in_array($logTarget, ['script', 'db', 'both'], true) ? $logTarget : 'both';
    $safeVal   = str_replace(['"', ';', "\r", "\n"], '', trim($validity)) ?: '1d';
    $safePro   = str_replace(['"', ';', "\r", "\n"], '', trim($mtProfile));

    $recordCmd = '';
    if (in_array($expMode, ['remc', 'ntfc'], true)) {
        $recordParts = [
            ':local time [/system clock get time];',
            ':local date [/system clock get date];',
            ':local year [:pick $date 0 4];',
            ':local month [:pick $date 5 7];',
            ':local mac $"mac-address";',
        ];
        if ($logTarget === 'script' || $logTarget === 'both') {
            $recordParts[] = ':local scriptname "$date-|-$time-|-$user-|-' . $netPrice . '-|-$address-|-$mac-|-' . $safeVal . '-|-' . $safePro . '-|-$comment";';
            $recordParts[] = ':local owner "$month$year";';
            $recordParts[] = ':do { /system script add name=$scriptname owner=$owner source=$date comment="mikhmon"; } on-error={};';
        }
        if (($logTarget === 'db' || $logTarget === 'both') && $ingestUrl !== '' && $ingestToken !== '') {
            $safeUrl = str_replace(['"', "\r", "\n"], '', trim($ingestUrl));
            $safeTok = str_replace(['"', "\r", "\n"], '', trim($ingestToken));
            $recordParts[] = ':do { /tool fetch url=("' . $safeUrl . '?k=' . $safeTok . '&u=$user&p=' . $netPrice . '&r=' . $sellPrice . '&pr=' . $safePro . '&d=$date&t=$time&rid=' . max(0, $routerId) . '&c=" . $comment) keep-result=no; } on-error={};';
        }
        $recordCmd = implode('', $recordParts);
    }

    $expBlock = ':local comment [/ip hotspot user get [find where name=$user] comment];'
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
        . '/system scheduler remove [find where name=$user];';

    if ($autoBinding) {
        $qArgs = buildSimpleQueueArgs($rateLimit, $queueParent, $queueType);
        $qAdd  = '/queue simple add name=$qname comment=$interface target=$address' . ($qArgs !== '' ? ' ' . $qArgs : '') . ';';

        return ':put ",' . $expMode . ',' . $sellPrice . ',' . $safeVal . ',' . $netPrice . ',,' . $lockMac . ',";'
            . "\r\n" . $expBlock
            . "\r\n" . $recordCmd
            . '};'
            . "\r\n# === AUTO IP BINDING & KUNCI MAC ==="
            . "\r\n:local mac \$\"mac-address\";"
            . "\r\n:if ([:typeof \$mac] != \"nothing\" && \$mac != \"\" && \$mac != none) do={"
            . "\r\n  :if ([:len [/ip hotspot ip-binding find where mac-address=\$mac]] = 0) do={"
            . "\r\n    :do { /ip hotspot ip-binding add mac-address=\$mac type=bypassed comment=\$user; } on-error={};"
            . "\r\n  };"
            . "\r\n  :do { /ip hotspot user set mac-address=\$mac [find where name=\$user]; } on-error={};"
            . "\r\n};"
            . "\r\n# === PEMBUATAN / RESET SIMPLE QUEUE ==="
            . "\r\n:local qname \$user;"
            . "\r\n/queue simple remove [find where name=\$qname];"
            . "\r\n:do { " . $qAdd . " } on-error={};";
    }

    $lockCmd = ($lockMac === 'Enable')
        ? ':local mac $"mac-address"; /ip hotspot user set mac-address=$mac [find where name=$user];'
        : '';

    return ':put ",' . $expMode . ',' . $sellPrice . ',' . $safeVal . ',' . $netPrice . ',,' . $lockMac . ',";'
        . $expBlock
        . $lockCmd
        . $recordCmd
        . '};';
}

/**
 * Bangun script on-logout MikroTik aman untuk user Binding
 * (menjaga simple queue tetap ada bila user memiliki IP Binding bypassed).
 */
function buildHotspotOnLogoutBinding(
    string $rateLimit = '',
    string $queueParent = '4.HOTSPOT',
    string $queueType = 'hotspot cake/hotspot cake'
): string {
    $qArgs = buildSimpleQueueArgs($rateLimit, $queueParent, $queueType);
    $qAdd  = '/queue simple add name=$qname comment=$interface target=$address' . ($qArgs !== '' ? ' ' . $qArgs : '') . ';';

    return ":local qname \$user;\r\n"
        . ":local hasBinding false;\r\n"
        . ":foreach b in=[/ip hotspot ip-binding find where comment=\$user type=bypassed] do={\r\n"
        . "  :set hasBinding true;\r\n"
        . "};\r\n"
        . ":if (\$hasBinding = false) do={\r\n"
        . "  /queue simple remove [find name=\$qname];\r\n"
        . "  :do { " . $qAdd . " } on-error={};\r\n"
        . "};";
}

/**
 * Bangun script on-event /system/scheduler monitoring user expired
 * secara dinamis sesuai nama profile MikroTik.
 * Jika $autoBinding aktif: sinkron IP host ke Simple Queue (jika ada hanya
 * update target IP tanpa mengubah setting/counter lain; jika tidak ada otomatis dibuat).
 */
function buildHotspotMonitorScript(
    string $mtProfile,
    bool $autoBinding = false,
    string $rateLimit = '',
    string $queueParent = '4.HOTSPOT',
    string $queueType = 'hotspot cake/hotspot cake'
): string {
    $safePro = str_replace(['"', ';', "\r", "\n"], '', trim($mtProfile));

    if ($autoBinding) {
        $safeParent   = str_replace(['"', ';', "\r", "\n"], '', trim($queueParent));
        $parentFilter = ($safeParent !== '' && strtolower($safeParent) !== 'none')
            ? ' parent="' . $safeParent . '"'
            : '';
        $setParent    = ($safeParent !== '' && strtolower($safeParent) !== 'none')
            ? ' parent="' . $safeParent . '"'
            : '';
        $parentCheck  = ($safeParent !== '' && strtolower($safeParent) !== 'none')
            ? ' || ($curParent != "' . $safeParent . '")'
            : '';
        $qArgs = buildSimpleQueueArgs($rateLimit, $queueParent, $queueType);
        $qAdd  = '/queue simple add name=$uName target=$newTarget comment=$uName'
            . ($qArgs !== '' ? ' ' . $qArgs : '')
            . ' disabled=no;';

        return implode("\r\n", [
            ':local dateint do={',
            '    :local year [:pick $d 0 4];',
            '    :local month [:pick $d 5 7];',
            '    :local days [:pick $d 8 10];',
            '    :return [:tonum ($year . $month . $days)];',
            '};',
            ':local timeint do={',
            '    :local hours [:tonum [:pick $t 0 2]];',
            '    :local minutes [:tonum [:pick $t 3 5]];',
            '    :if ([:typeof $hours] != "num") do={ :set hours 0; };',
            '    :if ([:typeof $minutes] != "num") do={ :set minutes 0; };',
            '    :return (($hours * 60) + $minutes);',
            '};',
            ':local date [/system clock get date];',
            ':local time [/system clock get time];',
            ':local today [$dateint d=$date];',
            ':local curtime [$timeint t=$time];',
            ':foreach i in=[/ip hotspot user find where profile="' . $safePro . '"] do={',
            '    :local uComment [/ip hotspot user get $i comment];',
            '    :local uName    [/ip hotspot user get $i name];',
            '    :local userMac "";',
            '    :do { :set userMac [:tostr [/ip hotspot user get $i mac-address]]; } on-error={ :set userMac ""; };',
            '    :if ([:len $uComment] >= 16) do={',
            '        :if (([:pick $uComment 4 5] = "-") && ([:pick $uComment 7 8] = "-")) do={',
            '            :local gettime [:pick $uComment 11 16];',
            '            :local expd [$dateint d=$uComment];',
            '            :local expt [$timeint t=$gettime];',
            '            # CARI BINDING & HOST AKTIF TERBARU (anti-stale roaming)',
            '            :local bndId "";',
            '            :local fallbackBndId "";',
            '            :local bestHostId "";',
            '            :local bestIp "";',
            '            :local bestIdle 00:00:00;',
            '            :foreach b in=[/ip hotspot ip-binding find where type=bypassed disabled=no] do={',
            '                :local bComm "";',
            '                :local bMac "";',
            '                :do { :set bComm [:tostr [/ip hotspot ip-binding get $b comment]]; } on-error={ :set bComm ""; };',
            '                :do { :set bMac  [:tostr [/ip hotspot ip-binding get $b mac-address]]; } on-error={ :set bMac ""; };',
            '                :if (($bComm = "") && ($bMac != "")) do={',
            '                    :foreach h in=[/ip hotspot host find where mac-address=$bMac] do={',
            '                        :local hComm "";',
            '                        :do { :set hComm [:tostr [/ip hotspot host get $h comment]]; } on-error={ :set hComm ""; };',
            '                        :if ($hComm = $uName) do={',
            '                            :do { /ip hotspot ip-binding set $b comment=$uName; } on-error={};',
            '                            :set bComm $uName;',
            '                        };',
            '                    };',
            '                };',
            '                :local matched false;',
            '                :if ($bComm = $uName) do={ :set matched true; };',
            '                :if (($matched = false) && ($bComm = "") && ($userMac != "") && ($bMac = $userMac)) do={',
            '                    :set matched true;',
            '                };',
            '                :if ($matched = true) do={',
            '                    :if (($fallbackBndId = "") || ($bMac = $userMac)) do={ :set fallbackBndId $b; };',
            '                    :if ($bMac != "") do={',
            '                        :foreach h in=[/ip hotspot host find where mac-address=$bMac] do={',
            '                            :local hIp "";',
            '                            :do { :set hIp [:tostr [/ip hotspot host get $h to-address]]; } on-error={ :set hIp ""; };',
            '                            :if (($hIp = "") || ($hIp = "0.0.0.0")) do={',
            '                                :do { :set hIp [:tostr [/ip hotspot host get $h address]]; } on-error={ :set hIp ""; };',
            '                            };',
            '                            :local slashPos [:find $hIp "/"];',
            '                            :if ([:typeof $slashPos] = "num") do={ :set hIp [:pick $hIp 0 $slashPos]; };',
            '                            :if (($hIp != "") && ($hIp != "0.0.0.0")) do={',
            '                                :local hIdle 00:00:00;',
            '                                :do { :set hIdle [/ip hotspot host get $h idle-time]; } on-error={ :set hIdle 24855d00:00:00; };',
            '                                :local isBetter false;',
            '                                :if ($bestIp = "") do={',
            '                                    :set isBetter true;',
            '                                } else={',
            '                                    :if ($hIdle < $bestIdle) do={ :set isBetter true; };',
            '                                };',
            '                                :if ($isBetter = true) do={',
            '                                    :set bestIdle $hIdle;',
            '                                    :set bestIp $hIp;',
            '                                    :set bestHostId $h;',
            '                                    :set bndId $b;',
            '                                };',
            '                            };',
            '                        };',
            '                    };',
            '                };',
            '            };',
            '            :if ($bndId = "") do={ :set bndId $fallbackBndId; };',
            '            :if ($bestHostId != "") do={',
            '                :local hComm "";',
            '                :do { :set hComm [:tostr [/ip hotspot host get $bestHostId comment]]; } on-error={ :set hComm ""; };',
            '                :if ($hComm = "") do={ :do { /ip hotspot host set $bestHostId comment=$uName; } on-error={}; };',
            '            };',
            '            :local expired false;',
            '            :if ($expd < $today) do={ :set expired true; };',
            '            :if (($expd = $today) && ($expt < $curtime)) do={ :set expired true; };',
            '            :local nowExpire false;',
            '            :if (($expd = $today) && ($expt = $curtime)) do={ :set nowExpire true; };',
            '            :if (($nowExpire = true) || ($expired = true)) do={',
            '                :foreach a in=[/ip hotspot active find where user=$uName] do={ :do { /ip hotspot active remove $a; } on-error={}; };',
            '                :foreach b in=[/ip hotspot ip-binding find where comment=$uName] do={ :do { /ip hotspot ip-binding remove $b; } on-error={}; };',
            '                :foreach q in=[/queue simple find where name=$uName' . $parentFilter . ' dynamic=no] do={',
            '                    :do {',
            '                        :log warning ("' . $safePro . ': Hapus Queue (Expired): " . $uName);',
            '                        /queue simple remove $q;',
            '                    } on-error={};',
            '                };',
            '                :do { /ip hotspot user remove $i; } on-error={};',
            '            } else={',
            '                :if (($bndId != "") && ($bestIp != "")) do={',
            '                    :local newTarget ($bestIp . "/32");',
            '                    :local queId "";',
            '                    :foreach q in=[/queue simple find where name=$uName' . $parentFilter . '] do={',
            '                        :local isDyn false;',
            '                        :do { :set isDyn [/queue simple get $q dynamic]; } on-error={ :set isDyn true; };',
            '                        :if (($isDyn = false) && ($queId = "")) do={ :set queId $q; };',
            '                    };',
            '                    :if ($queId = "") do={',
            '                        :foreach q in=[/queue simple find where name=$uName] do={',
            '                            :local isDyn false;',
            '                            :local qPar "";',
            '                            :do { :set isDyn [/queue simple get $q dynamic]; } on-error={ :set isDyn true; };',
            '                            :do { :set qPar [:tostr [/queue simple get $q parent]]; } on-error={ :set qPar ""; };',
            '                            :if (($isDyn = false) && ($qPar != "3.PPPOE-STATIC") && ($queId = "")) do={ :set queId $q; };',
            '                        };',
            '                    };',
            '                    :if ($queId = "") do={',
            '                        :do {',
            '                            ' . $qAdd,
            '                            :log warning ("' . $safePro . ': Add Queue " . $uName . " target=" . $newTarget);',
            '                        } on-error={',
            '                            :log error ("' . $safePro . ': Gagal add queue " . $uName . " target=" . $newTarget);',
            '                        };',
            '                    } else={',
            '                        :local qValid true;',
            '                        :local curTarget "";',
            '                        :local curParent "";',
            '                        :local curDisabled false;',
            '                        :do {',
            '                            :local rawTarget [/queue simple get $queId target];',
            '                            :set curTarget [:tostr ($rawTarget->0)];',
            '                            :if ([:len $curTarget] = 0) do={ :set curTarget [:tostr $rawTarget]; };',
            '                            :set curParent [:tostr [/queue simple get $queId parent]];',
            '                            :set curDisabled [/queue simple get $queId disabled];',
            '                        } on-error={ :set qValid false; };',
            '                        :if ($qValid = true) do={',
            '                            :if (($curTarget != $newTarget)' . $parentCheck . ' || ($curDisabled = true)) do={',
            '                                :do {',
            '                                    /queue simple set $queId target=$newTarget' . $setParent . ' disabled=no;',
            '                                    :log warning ("' . $safePro . ': Set Queue " . $uName . " " . $curTarget . " -> " . $newTarget);',
            '                                } on-error={',
            '                                    :log error ("' . $safePro . ': Gagal set queue " . $uName . " target=" . $newTarget);',
            '                                };',
            '                            };',
            '                        };',
            '                    };',
            '                };',
            '            };',
            '        };',
            '    };',
            '};',
        ]);
    }

    return implode("\r\n", [
        ':local dateint do={',
        '    :local year [:pick $d 0 4];',
        '    :local month [:pick $d 5 7];',
        '    :local days [:pick $d 8 10];',
        '    :return [:tonum ($year . $month . $days)];',
        '};',
        ':local timeint do={',
        '    :local hours [:tonum [:pick $t 0 2]];',
        '    :local minutes [:tonum [:pick $t 3 5]];',
        '    :if ([:typeof $hours] != "num") do={ :set hours 0; };',
        '    :if ([:typeof $minutes] != "num") do={ :set minutes 0; };',
        '    :return (($hours * 60) + $minutes);',
        '};',
        ':local date [/system clock get date];',
        ':local time [/system clock get time];',
        ':local today [$dateint d=$date];',
        ':local curtime [$timeint t=$time];',
        ':foreach i in=[/ip hotspot user find where profile="' . $safePro . '"] do={',
        '    :local uComment [/ip hotspot user get $i comment];',
        '    :local uName    [/ip hotspot user get $i name];',
        '    :if ([:len $uComment] >= 16) do={',
        '        :if (([:pick $uComment 4 5] = "-") && ([:pick $uComment 7 8] = "-")) do={',
        '            :local gettime [:pick $uComment 11 16];',
        '            :local expd [$dateint d=$uComment];',
        '            :local expt [$timeint t=$gettime];',
        '            :local isExpired false;',
        '            :if ($expd < $today) do={ :set isExpired true; };',
        '            :if (($expd = $today) && ($expt <= $curtime)) do={ :set isExpired true; };',
        '            :if ($isExpired = true) do={',
        '                :log warning ("' . $safePro . ': Expired user " . $uName);',
        '                :foreach a in=[/ip hotspot active find where user=$uName] do={ :do { /ip hotspot active remove $a; } on-error={}; };',
        '                :do { /ip hotspot user remove $i; } on-error={};',
        '            };',
        '        };',
        '    };',
        '};',
    ]);
}

function parseHotspotOnLoginMeta(string $onLogin, string $onLogout = ''): array
{
    $hasScript = stripos($onLogin, '/system script add') !== false;
    $hasDb     = stripos($onLogin, 'income_log.php') !== false;
    $logTarget = ($hasScript && $hasDb) ? 'both' : ($hasDb ? 'db' : ($hasScript ? 'script' : incomeStorageMode()));

    $meta = [
        'has_onlogin'  => trim($onLogin) !== '',
        'has_onlogout' => trim($onLogout) !== '',
        'auto_binding' => stripos($onLogin, '/ip hotspot ip-binding add') !== false,
        'log_target'   => $logTarget,
        'exp_mode'     => 'remc',
        'lock_mac'     => 'Enable',
        'queue_parent' => '4.HOTSPOT',
        'queue_type'   => 'hotspot cake/hotspot cake',
        'queue_rate'   => '',
    ];
    if (preg_match('/:put\s*\(?\s*",([^,"]*),([^,"]*),([^,"]*),([^,"]*),([^,"]*),([^,"]*),"\)?/', $onLogin, $m)) {
        $em = strtolower(trim($m[1]));
        if (in_array($em, ['remc', 'rem', 'ntfc', 'ntf', '0'], true)) {
            $meta['exp_mode'] = $em;
        }
        $lm = ucfirst(strtolower(trim($m[6])));
        if (in_array($lm, ['Enable', 'Disable'], true)) {
            $meta['lock_mac'] = $lm;
        }
    }
    if ($meta['auto_binding']) {
        if (preg_match('/\/queue\s+simple\s+add\b([^;]+)/i', $onLogin, $qm)) {
            $qLine = $qm[1];
            if (preg_match('/parent="([^"]*)"/i', $qLine, $pm)) {
                $meta['queue_parent'] = trim($pm[1]);
            }
            if (preg_match('/queue="([^"]*)"/i', $qLine, $tm)) {
                $meta['queue_type'] = trim($tm[1]);
            }
            $rlParts = [];
            foreach (['max-limit', 'burst-limit', 'burst-threshold', 'burst-time', 'priority', 'limit-at'] as $k) {
                if (preg_match('/' . preg_quote($k, '/') . '="([^"]*)"/i', $qLine, $km)) {
                    $rlParts[$k] = trim($km[1]);
                }
            }
            if (!empty($rlParts['max-limit'])) {
                $meta['queue_rate'] = trim(implode(' ', array_filter([
                    $rlParts['max-limit'] ?? '',
                    $rlParts['burst-limit'] ?? '',
                    $rlParts['burst-threshold'] ?? '',
                    $rlParts['burst-time'] ?? '',
                    $rlParts['priority'] ?? '',
                    $rlParts['limit-at'] ?? '',
                ], static fn($v) => $v !== '')));
            }
        }
    }
    return $meta;
}

function assertMtOk(mixed $res, string $context): void
{
    if (!is_array($res)) {
        return;
    }
    if (!empty($res['!trap'][0]['message'])) {
        throw new RuntimeException($context . ': ' . (string) $res['!trap'][0]['message']);
    }
    if (!empty($res['!fatal'][0]['message'])) {
        throw new RuntimeException($context . ': ' . (string) $res['!fatal'][0]['message']);
    }
}

/**
 * Cari scheduler monitoring yang terkait dengan suatu profile MikroTik.
 * Mengecek urutan: nama persis $mtProfile (seperti BINDING / 1-BULAN),
 * MON-$mtProfile, comment=MON-$mtProfile, comment=Monitor Profile $mtProfile.
 */
function findHotspotScheduler(RouterosAPI $api, string $mtProfile): array
{
    $schName = 'MON-' . $mtProfile;
    $queries = [
        ['?name' => $mtProfile],
        ['?name' => $schName],
        ['?comment' => $schName],
        ['?comment' => 'Monitor Profile ' . $mtProfile],
    ];
    foreach ($queries as $q) {
        $found = $api->comm('/system/scheduler/print', $q);
        if (is_array($found) && !empty($found[0]['.id'])) {
            return $found[0];
        }
    }
    return [];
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
        $autoBinding = !empty($_POST['auto_binding']);
        $logTarget   = strtolower(trim((string) ($_POST['log_target'] ?? incomeStorageMode())));
        if (!in_array($logTarget, ['script', 'db', 'both'], true)) {
            $logTarget = 'both';
        }
        $queueParent = trim((string) ($_POST['queue_parent'] ?? '4.HOTSPOT')) ?: '4.HOTSPOT';
        $queueType   = trim((string) ($_POST['queue_type'] ?? 'hotspot cake/hotspot cake')) ?: 'hotspot cake/hotspot cake';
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
                    if ($autoBinding) {
                        // Mode Binding menggunakan Simple Queue manual (tanpa dynamic rate-limit profile)
                        $mtParams['rate-limit'] = '';
                    } elseif ($rateLimit !== '') {
                        $mtParams['rate-limit'] = $rateLimit;
                    }
                    if ($writeScript && strtolower($mtProfile) !== 'default') {
                        if ($expMode === '0') {
                            $mtParams['on-login']  = '';
                            $mtParams['on-logout'] = '';
                        } else {
                            $netPrice = ($margin > 0) ? $margin : $amount;
                            $scheme   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                            $baseOrigin = (defined('ALLOWED_ORIGIN') && trim((string) ALLOWED_ORIGIN) !== '')
                                ? rtrim(trim((string) ALLOWED_ORIGIN), '/')
                                : ($scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
                            $ingestUrl   = $baseOrigin . '/simple/api/income_log.php';
                            $ingestToken = ($logTarget === 'db' || $logTarget === 'both') ? incomeLogIngestToken($pdo) : '';
                            $activeRid   = defined('ROUTER_ID') ? (int) ROUTER_ID : 0;

                            $mtParams['on-login'] = buildHotspotOnLogin(
                                $mtProfile,
                                $amount,
                                $netPrice,
                                $validity,
                                $expMode,
                                $lockMac,
                                $autoBinding,
                                $rateLimit,
                                $queueParent,
                                $queueType,
                                $logTarget,
                                $ingestUrl,
                                $ingestToken,
                                $activeRid
                            );
                            $mtParams['on-logout'] = $autoBinding
                                ? buildHotspotOnLogoutBinding($rateLimit, $queueParent, $queueType)
                                : '';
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
                        $resProf = $api->comm('/ip/hotspot/user/profile/set', $mtParams);
                        assertMtOk($resProf, 'Gagal update profile MikroTik');
                    } else {
                        $resProf = $api->comm('/ip/hotspot/user/profile/add', $mtParams);
                        assertMtOk($resProf, 'Gagal tambah profile MikroTik');
                    }

                    // Sinkron System Scheduler monitoring (mendukung nama $profile seperti BINDING/1-BULAN maupun MON-$profile)
                    $schLabel = $autoBinding ? $mtProfile : ('MON-' . $mtProfile);
                    if ($writeScript && strtolower($mtProfile) !== 'default') {
                        $existingSch = findHotspotScheduler($api, $mtProfile);
                        $schId       = (string) ($existingSch['.id'] ?? '');
                        $schName     = !empty($existingSch['name']) ? (string) $existingSch['name'] : $schLabel;

                        if ($expMode === '0') {
                            if ($schId !== '') {
                                $resSch = $api->comm('/system/scheduler/remove', ['.id' => $schId]);
                                assertMtOk($resSch, 'Gagal hapus scheduler MikroTik');
                            }
                        } else {
                            $schParams = [
                                'name'       => $schName,
                                'comment'    => $autoBinding ? ('Monitor Profile ' . $mtProfile) : ('MON-' . $mtProfile),
                                'start-time' => $autoBinding ? 'startup' : '00:01:00',
                                'interval'   => $autoBinding ? '00:00:30' : '00:05:00',
                                'on-event'   => buildHotspotMonitorScript(
                                    $mtProfile,
                                    $autoBinding,
                                    $rateLimit,
                                    $queueParent,
                                    $queueType
                                ),
                            ];
                            if ($schId !== '') {
                                // Jangan ubah start-time jika scheduler sudah ada
                                unset($schParams['start-time']);
                                $schParams['.id'] = $schId;
                                $resSch = $api->comm('/system/scheduler/set', $schParams);
                                assertMtOk($resSch, 'Gagal update scheduler MikroTik');
                            } else {
                                $resSch = $api->comm('/system/scheduler/add', $schParams);
                                assertMtOk($resSch, 'Gagal tambah scheduler MikroTik');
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
                    $extraMsg = '';
                    if ($writeScript && $expMode !== '0' && strtolower($mtProfile) !== 'default') {
                        $extraMsg = $autoBinding
                            ? " (+ binding on-login/on-logout & scheduler {$schName})."
                            : " (+ on-login & scheduler {$schName}).";
                    }
                    $successMessage = "Profil \"{$dispName}\" ({$mtProfile}) berhasil disimpan ke Database & MikroTik" . ($extraMsg !== '' ? $extraMsg : '.');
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
                            $existingSch = findHotspotScheduler($api, $mtName);
                            if (!empty($existingSch['.id'])) {
                                $api->comm('/system/scheduler/remove', ['.id' => (string) $existingSch['.id']]);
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
        '.proplist' => '.id,name,rate-limit,address-pool,shared-users,session-timeout,on-login,on-logout',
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
    $onLogMeta = parseHotspotOnLoginMeta((string) ($mt['on-login'] ?? ''), (string) ($mt['on-logout'] ?? ''));
    $schObj    = $mtSchedulers[$profName]
        ?? $mtSchedulers['MON-' . $profName]
        ?? $mtSchedulers['Monitor Profile ' . $profName]
        ?? null;
    $hasSch    = is_array($schObj);
    $schName   = $hasSch ? (string) ($schObj['name'] ?? ('MON-' . $profName)) : '';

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
        'rate_limit'     => trim((string) ($mt['rate-limit'] ?? '')) ?: (trim((string) ($db['p_simple'] ?? '')) ?: $onLogMeta['queue_rate']),
        'address_pool'   => trim((string) ($mt['address-pool'] ?? 'none')) ?: 'none',
        'shared_users'   => (int) ($mt['shared-users'] ?? 1) ?: 1,
        'has_onlogin'    => $onLogMeta['has_onlogin'],
        'has_onlogout'   => $onLogMeta['has_onlogout'],
        'auto_binding'   => $onLogMeta['auto_binding'],
        'log_target'     => $onLogMeta['log_target'],
        'queue_parent'   => $onLogMeta['queue_parent'],
        'queue_type'     => $onLogMeta['queue_type'],
        'has_scheduler'  => $hasSch,
        'sch_name'       => $schName,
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
                                    <?php if (!empty($p['auto_binding'])): ?>
                                        <span class="sync-pill synced" title="Auto IP Binding (comment=user) &amp; Simple Queue (name=user)">🔗 Binding</span>
                                    <?php endif; ?>
                                    <?php if (!empty($p['has_onlogin'])):
                                        $ltLbl = match ($p['log_target'] ?? 'script') {
                                            'both'  => '💾 DB+Script',
                                            'db'    => '💾 DB',
                                            default => '📜 Script',
                                        };
                                    ?>
                                        <span class="sync-pill synced" title="Script on-login aktif (<?= hsEsc($p['exp_mode']) ?> · MAC <?= hsEsc($p['lock_mac']) ?> · Log <?= hsEsc($p['log_target'] ?? 'script') ?>)">⚡ On-Login</span>
                                        <span class="sync-pill synced" title="Tujuan pencatatan pendapatan: <?= hsEsc($p['log_target'] ?? 'script') ?>"><?= $ltLbl ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($p['has_scheduler'])): ?>
                                        <span class="sync-pill synced" title="System Scheduler monitoring aktif (<?= hsEsc($p['sch_name']) ?>)">⏱ <?= hsEsc($p['sch_name']) ?></span>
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
                        <input type="number" name="p_price" id="f_price" class="form-control" min="0" step="1" value="0" required>
                    </div>
                    <div class="col-6 form-group">
                        <label for="f_margin">Harga Modal Seller (Rp)</label>
                        <input type="number" name="p_margin" id="f_margin" class="form-control" min="0" step="1" value="0">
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

                    <div class="col-4 form-group mb-2">
                        <label for="f_expmode">Expired Mode</label>
                        <select name="exp_mode" id="f_expmode" class="form-control">
                            <option value="remc">remc — Remove &amp; Record</option>
                            <option value="rem">rem — Remove Only</option>
                            <option value="ntfc">ntfc — Notice &amp; Record</option>
                            <option value="ntf">ntf — Notice Only</option>
                            <option value="0">0 — Tanpa Script</option>
                        </select>
                    </div>
                    <div class="col-4 form-group mb-2">
                        <label for="f_log_target">Simpan Log Pendapatan</label>
                        <select name="log_target" id="f_log_target" class="form-control">
                            <option value="both" <?= incomeStorageMode($pdo) === 'both' ? 'selected' : '' ?>>Keduanya (Script + DB)</option>
                            <option value="script" <?= incomeStorageMode($pdo) === 'script' ? 'selected' : '' ?>>System Script Saja</option>
                            <option value="db" <?= incomeStorageMode($pdo) === 'db' ? 'selected' : '' ?>>Database SQLite Saja</option>
                        </select>
                    </div>
                    <div class="col-4 form-group mb-2">
                        <label for="f_lockmac">Lock MAC Address</label>
                        <select name="lock_mac" id="f_lockmac" class="form-control">
                            <option value="Enable">Enable (1 Perangkat)</option>
                            <option value="Disable">Disable (Bebas Ganti)</option>
                        </select>
                    </div>
                    <div class="col-12 form-group mb-2">
                        <div class="custom-control custom-checkbox">
                            <input type="checkbox" class="custom-control-input" id="f_auto_binding" name="auto_binding" value="1">
                            <label class="custom-control-label font-weight-bold" for="f_auto_binding" style="font-size:.82rem;">
                                🔗 Aktifkan Opsi Binding (Auto IP Binding <code>comment=$user</code> &amp; Simple Queue <code>name=$user</code>)
                            </label>
                        </div>
                    </div>
                    <div class="col-12" id="bindingQueueWrap" style="display:none;">
                        <div class="form-row">
                            <div class="col-6 form-group mb-2">
                                <label for="f_queue_parent">Parent Queue</label>
                                <input type="text" name="queue_parent" id="f_queue_parent" class="form-control" value="4.HOTSPOT" placeholder="4.HOTSPOT">
                            </div>
                            <div class="col-6 form-group mb-2">
                                <label for="f_queue_type">Queue Type</label>
                                <input type="text" name="queue_type" id="f_queue_type" class="form-control" value="hotspot cake/hotspot cake" placeholder="hotspot cake/hotspot cake">
                            </div>
                        </div>
                    </div>
                    <div class="col-12 form-group mb-0">
                        <div class="custom-control custom-checkbox mb-1">
                            <input type="checkbox" class="custom-control-input" id="f_write_onlogin" name="write_onlogin" value="1" checked>
                            <label class="custom-control-label" for="f_write_onlogin" style="font-size:.78rem;">
                                Tulis script <code>on-login</code> / <code>on-logout</code> &amp; system scheduler dinamis ke MikroTik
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
