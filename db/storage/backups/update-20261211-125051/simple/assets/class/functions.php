<?php
function formatUptime($uptime) {
    $uptime = str_replace(' ', '', $uptime);
    $weeks = $days = $hours = $minutes = 0;
    if (preg_match('/(\d+)w/', $uptime, $w)) $weeks = (int)$w[1];
    if (preg_match('/(\d+)d/', $uptime, $d)) $days = (int)$d[1];
    if (preg_match('/(\d+)h/', $uptime, $h)) $hours = (int)$h[1];
    if (preg_match('/(\d+)m/', $uptime, $m)) $minutes = (int)$m[1];
    $totalDays = ($weeks * 7) + $days;
    return sprintf('%d Day : %02d Hour : %02d Minute', $totalDays, $hours, $minutes);
}
?>